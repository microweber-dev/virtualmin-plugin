<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

use function Laravel\Prompts\password as promptPassword;
use function Laravel\Prompts\text as promptText;

/**
 * Creates (or resets the password of) a Filament admin user.
 *
 * Filament ships its own `make:filament-user` but it is strictly
 * interactive (Laravel Prompts), which fails the moment an operator
 * runs the install over Ansible / Terraform `remote-exec` / a CI
 * runner. This command is the orchestrator-friendly companion: same
 * outcome, but accepts every input as a flag, generates a random
 * password when one isn't supplied, and idempotently resets the
 * password when re-run with the same email.
 *
 *   sudo -u root php artisan mw:make-admin                                # interactive
 *   sudo -u root php artisan mw:make-admin --email=a@b.c --password=...   # non-interactive
 *   sudo -u root php artisan mw:make-admin --email=a@b.c                  # auto-gen pw
 */
class MakeAdmin extends Command
{
    protected $signature = 'mw:make-admin
        {--name= : Display name (default: "Admin")}
        {--email= : Login email (required when --no-interaction)}
        {--password= : Plain password (omit to auto-generate a 16-char one and print it)}';

    protected $description = 'Create or reset a Filament admin user for the dashboard';

    public function handle(): int
    {
        // `--no-interaction` is the Symfony global flag that orchestrators
        // (and our test suite) pass to suppress prompts. Anything else
        // means a human is at the terminal.
        $interactive = ! ($this->option('no-interaction') === true || $this->input->getOption('no-interaction') === true);

        $name = (string) ($this->option('name') ?? '');
        if ($name === '') {
            $name = $interactive ? promptText('Name', default: 'Admin') : 'Admin';
        }

        $email = (string) ($this->option('email') ?? '');
        if ($email === '') {
            if (! $interactive) {
                $this->error('--email is required in non-interactive mode');
                return self::FAILURE;
            }
            $email = promptText('Email', required: true, validate: fn ($v) => filter_var($v, FILTER_VALIDATE_EMAIL) ? null : 'Must be a valid email');
        }

        $password = (string) ($this->option('password') ?? '');
        $generated = false;
        if ($password === '') {
            if ($interactive) {
                $password = promptPassword('Password (leave blank to auto-generate)');
            }
            if ($password === '') {
                $password = Str::password(16, symbols: false);
                $generated = true;
            }
        }

        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => Hash::make($password)],
        );

        $this->info(($user->wasRecentlyCreated ? 'Created' : 'Updated') . " admin: {$user->email} (id={$user->id})");
        if ($generated) {
            $this->line('');
            $this->warn("Generated password: {$password}");
            $this->line('Store it now — it is not echoed again.');
        }

        return self::SUCCESS;
    }
}
