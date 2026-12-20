<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|rateLimit|127.0.0.1'));
        RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));

        parent::tearDown();
    }

    public function test_repeated_failed_logins_return_429(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('secret-pass'),
        ]);

        $component = Livewire::test(Login::class);

        for ($attempt = 0; $attempt < Login::MAX_ATTEMPTS; $attempt++) {
            $component
                ->set('data.email', $user->email)
                ->set('data.password', 'wrong-pass')
                ->set('data.remember', false)
                ->call('authenticate');

            $this->assertGuest();
        }

        $component
            ->set('data.email', $user->email)
            ->set('data.password', 'secret-pass')
            ->set('data.remember', false)
            ->call('authenticate')
            ->assertStatus(429);

        $this->assertGuest();
    }
}
