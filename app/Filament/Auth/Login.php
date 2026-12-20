<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Notifications\Notification;

/**
 * Panel sign-in. Filament's stock page allows 5 attempts per minute.
 * This page caps that at 3 and answers the next attempt with HTTP 429
 * plus a lockout notice, so a script cannot keep guessing.
 */
class Login extends BaseLogin
{
    public const MAX_ATTEMPTS = 3;

    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null)
    {
        $maxAttempts = min((int) $maxAttempts, self::MAX_ATTEMPTS);

        try {
            parent::rateLimit($maxAttempts, $decaySeconds, $method, $component);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            abort(429, 'Too many login attempts. Try again in '.$exception->secondsUntilAvailable.' seconds.');
        }
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        $seconds = max(1, (int) $exception->secondsUntilAvailable);

        return Notification::make()
            ->title('Too many login attempts')
            ->body("This sign-in is locked for {$seconds} seconds. Wait, then try again.")
            ->danger();
    }
}
