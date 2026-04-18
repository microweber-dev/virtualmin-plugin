<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Pins the `mw:make-admin` artisan command. Operators discover this
 * command through the install summary; if it ever stops creating a
 * usable admin user, every fresh install effectively can't log in.
 */
class MakeAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_new_admin_user_with_the_supplied_password(): void
    {
        $this->artisan('mw:make-admin', [
            '--email' => 'ops@example.com',
            '--password' => 'sup3r-s3cret!',
            '--name' => 'Ops',
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('Created admin: ops@example.com')
            ->assertExitCode(0);

        $user = User::where('email', 'ops@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('Ops', $user->name);
        $this->assertTrue(Hash::check('sup3r-s3cret!', $user->password));
        $this->assertTrue(Auth::attempt(['email' => 'ops@example.com', 'password' => 'sup3r-s3cret!']));
    }

    public function test_re_running_with_the_same_email_resets_the_password(): void
    {
        User::create([
            'name' => 'Old',
            'email' => 'admin@example.com',
            'password' => Hash::make('old-pw'),
        ]);

        $this->artisan('mw:make-admin', [
            '--email' => 'admin@example.com',
            '--password' => 'new-pw',
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('Updated admin: admin@example.com')
            ->assertExitCode(0);

        $this->assertTrue(Auth::attempt(['email' => 'admin@example.com', 'password' => 'new-pw']));
        $this->assertFalse(Auth::attempt(['email' => 'admin@example.com', 'password' => 'old-pw']));
        $this->assertSame(1, User::where('email', 'admin@example.com')->count());
    }

    public function test_generates_and_prints_a_password_when_none_is_supplied(): void
    {
        $this->artisan('mw:make-admin', ['--email' => 'auto@example.com', '--no-interaction' => true])
            ->expectsOutputToContain('Generated password:')
            ->assertExitCode(0);

        $this->assertTrue(User::where('email', 'auto@example.com')->exists());
    }

    public function test_errors_when_email_missing_in_non_interactive_mode(): void
    {
        $this->artisan('mw:make-admin', ['--no-interaction' => true])
            ->expectsOutputToContain('--email is required in non-interactive mode')
            ->assertExitCode(1);
    }
}
