<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filament\Clusters\Microweber\Pages\PhpManager;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Tests\TestCase;

class PhpManagerTest extends TestCase
{
    // ----------------------------------------------------------------
    // PhpManager::parseIni — pure helper
    // ----------------------------------------------------------------

    public function test_parse_ini_handles_basic_pairs(): void
    {
        $out = PhpManager::parseIni("memory_limit = 256M\nupload_max_filesize = 64M");
        $this->assertSame(['memory_limit' => '256M', 'upload_max_filesize' => '64M'], $out);
    }

    public function test_parse_ini_skips_comments_and_blanks(): void
    {
        $out = PhpManager::parseIni("# comment\n\n; semicolon-comment\nmemory_limit = 128M\n");
        $this->assertSame(['memory_limit' => '128M'], $out);
    }

    public function test_parse_ini_skips_lines_without_equals(): void
    {
        $out = PhpManager::parseIni("garbage line\nmemory_limit = 64M");
        $this->assertSame(['memory_limit' => '64M'], $out);
    }

    public function test_parse_ini_skips_empty_values(): void
    {
        // Empty value would set the directive to empty string —
        // operators almost never want that, and modify-php-ini
        // doesn't have a "remove" subcommand we can use here, so
        // the page's contract is "leave it alone if empty".
        $out = PhpManager::parseIni("post_max_size = \nmemory_limit = 256M");
        $this->assertSame(['memory_limit' => '256M'], $out);
    }

    public function test_parse_ini_preserves_value_with_equals_or_spaces(): void
    {
        $out = PhpManager::parseIni('error_log = /var/log/php_errors=mw.log');
        $this->assertSame(['error_log' => '/var/log/php_errors=mw.log'], $out);
    }

    public function test_render_ini_sorts_keys_for_stable_diffs(): void
    {
        $rendered = PhpManager::renderIni([
            'upload_max_filesize' => '64M',
            'memory_limit'        => '256M',
        ]);
        // Sorted alphabetically so re-saves produce stable diffs.
        $this->assertSame("memory_limit = 256M\nupload_max_filesize = 64M", $rendered);
    }

    public function test_render_ini_returns_empty_string_for_empty_map(): void
    {
        $this->assertSame('', PhpManager::renderIni([]));
    }

    public function test_parse_ini_round_trips_through_render_ini(): void
    {
        $original = ['memory_limit' => '256M', 'post_max_size' => '32M'];
        $rendered = PhpManager::renderIni($original);
        $parsed   = PhpManager::parseIni($rendered);
        $this->assertSame($original, $parsed);
    }

    // ----------------------------------------------------------------
    // VirtualminCliService::setPhpMode + setPhpIni + listPhpIni
    // ----------------------------------------------------------------

    public function test_set_php_mode_invokes_modify_web_with_mode_flag(): void
    {
        Process::fake([
            '*' => Process::result(output: 'OK', exitCode: 0),
        ]);

        $r = (new VirtualminCliService())->setPhpMode('site.test', 'fcgid');

        $this->assertSame('success', $r['status']);
        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;
            return str_contains($cmd, 'modify-web')
                && str_contains($cmd, "'site.test'")
                && str_contains($cmd, '--mode')
                && str_contains($cmd, "'fcgid'");
        });
    }

    public function test_set_php_mode_returns_error_on_non_zero_exit(): void
    {
        Process::fake([
            // The CLI service's $result->failed() check throws via the
            // Log::error path; result envelope construction itself
            // reads exit_code so any non-zero is a fail. Use exitCode=1
            // and assert the envelope shape — error string capture
            // depends on whether the underlying fake propagates
            // errorOutput. Either way 'error' status is the contract.
            '*' => Process::result(output: 'unknown mode', exitCode: 1),
        ]);

        try {
            $r = (new VirtualminCliService())->setPhpMode('site.test', 'bogus');
        } catch (\RuntimeException $e) {
            // execute() wraps non-zero exits in RuntimeException
            // for sanity-check verbs. setPhpMode goes through
            // executeRawAsArray which DOES NOT throw — but execute()
            // does call Log::error before returning, regardless.
            $this->fail('setPhpMode should not throw: ' . $e->getMessage());
        }
        $this->assertSame('error', $r['status']);
    }

    public function test_set_php_ini_throws_on_empty_values(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('setPhpIni: $values must not be empty');

        (new VirtualminCliService())->setPhpIni('site.test', []);
    }

    public function test_set_php_ini_emits_repeated_ini_name_and_ini_value_flags(): void
    {
        Process::fake([
            '*' => Process::result(output: 'Set 2 values', exitCode: 0),
        ]);

        $r = (new VirtualminCliService())->setPhpIni('site.test', [
            'memory_limit'        => '256M',
            'upload_max_filesize' => '64M',
        ]);

        $this->assertSame('success', $r['status']);

        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            // Each --ini-name + --ini-value pair should appear twice
            // because buildArgs expands the array values into repeated
            // flags. We don't compare exact counts in the string form
            // (substr_count is fine) — we just need to see both keys
            // and both values present.
            $iniNameCount  = substr_count($cmd, '--ini-name');
            $iniValueCount = substr_count($cmd, '--ini-value');

            return str_contains($cmd, 'modify-php-ini')
                && $iniNameCount === 2
                && $iniValueCount === 2
                && str_contains($cmd, "'memory_limit'")
                && str_contains($cmd, "'256M'")
                && str_contains($cmd, "'upload_max_filesize'")
                && str_contains($cmd, "'64M'");
        });
    }

    public function test_list_php_ini_parses_multiline_output(): void
    {
        Process::fake([
            '*' => Process::result(
                output:
                    "memory_limit: 256M\n" .
                    "post_max_size: 32M\n" .
                    "upload_max_filesize: 64M\n",
                exitCode: 0,
            ),
        ]);

        $out = (new VirtualminCliService())->listPhpIni('site.test', [
            'memory_limit', 'post_max_size', 'upload_max_filesize',
        ]);

        $this->assertSame([
            'memory_limit'        => '256M',
            'post_max_size'       => '32M',
            'upload_max_filesize' => '64M',
        ], $out);
    }

    public function test_list_php_ini_returns_empty_array_on_empty_names_argument(): void
    {
        // Vendor CLI requires --ini-name; we short-circuit empty
        // names without spawning a process to avoid the "must be
        // given at least once" upstream error.
        $this->assertSame(
            [],
            (new VirtualminCliService())->listPhpIni('site.test', []),
        );
    }

    public function test_list_php_ini_returns_empty_array_on_empty_output(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);
        $this->assertSame(
            [],
            (new VirtualminCliService())->listPhpIni('site.test', ['memory_limit']),
        );
    }

    public function test_list_php_ini_skips_lines_without_colon_and_comments(): void
    {
        Process::fake([
            '*' => Process::result(
                output: "# header\nmemory_limit: 128M\nbroken-line-no-colon\n",
                exitCode: 0,
            ),
        ]);

        $this->assertSame(
            ['memory_limit' => '128M'],
            (new VirtualminCliService())->listPhpIni('site.test', ['memory_limit']),
        );
    }

    public function test_list_php_ini_emits_repeated_ini_name_flags(): void
    {
        Process::fake([
            '*' => Process::result(output: "memory_limit: 256M\npost_max_size: 32M\n", exitCode: 0),
        ]);

        (new VirtualminCliService())->listPhpIni('site.test', ['memory_limit', 'post_max_size']);

        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;
            return str_contains($cmd, 'list-php-ini')
                && substr_count($cmd, '--ini-name') === 2
                && str_contains($cmd, "'memory_limit'")
                && str_contains($cmd, "'post_max_size'");
        });
    }
}
