<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\MicroweberInstallation;
use App\Services\VirtualminCliService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Server overview stats panel.
 *
 * Surfaces four quick-glance numbers across the top of the dashboard:
 *
 *  - Total Virtualmin domains (from `virtualmin list-domains --name-only`)
 *  - Active Microweber installations
 *  - Disabled / errored MW installations (flagged when > 0)
 *  - Shared Microweber version (from /usr/share/microweber/latest/version.txt
 *    if present)
 *
 * The Virtualmin CLI call is cached for 60 s so rapid page revisits don't
 * fan out to `virtualmin list-domains` repeatedly. Anything that throws
 * on a half-provisioned host is swallowed and surfaced as "—" in the
 * stat value so the dashboard still loads.
 */
class ServerStatusWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'Server status';

    /**
     * Four stats. Filament's default for a count of 4 is four columns
     * from the @xl container (36rem), which clips the version card
     * once the sidebar is on screen. Stay at 1 then 2 until the
     * widget itself is @7xl (80rem / 1280px) wide.
     *
     * @var int | array<string, ?int> | null
     */
    protected int|array|null $columns = [
        'default' => 1,
        '@md' => 2,
        '@7xl' => 4,
    ];

    /**
     * Cache TTL for VirtualminCliService::listDomains() results.
     */
    protected const DOMAIN_CACHE_TTL = 60;

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $virtualmin = app(VirtualminCliService::class);

        $domains = $this->countDomains($virtualmin);
        $active = MicroweberInstallation::active()->count();
        $disabled = MicroweberInstallation::disabled()->count();
        $errored = MicroweberInstallation::errored()->count();
        $sharedVersion = $this->resolveSharedMicroweberVersion();

        $unhealthy = $disabled + $errored;

        return [
            Stat::make('Virtualmin domains', $domains ?? '—')
                ->description('Virtual servers known to Virtualmin')
                ->icon('heroicon-o-globe-alt')
                ->color($domains === null ? 'gray' : 'primary'),

            Stat::make('Microweber installs', (string) $active)
                ->description($active === 0 ? 'no active installations' : 'active installations')
                ->icon('heroicon-o-rocket-launch')
                ->color($active > 0 ? 'success' : 'gray'),

            Stat::make('Needs attention', (string) $unhealthy)
                ->description($this->unhealthyDescription($disabled, $errored))
                ->icon('heroicon-o-exclamation-triangle')
                ->color($unhealthy === 0 ? 'success' : ($errored > 0 ? 'danger' : 'warning')),

            Stat::make('Shared MW version', $sharedVersion ?? '—')
                ->description((string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest'))
                ->icon('heroicon-o-archive-box')
                ->color($sharedVersion === null ? 'gray' : 'primary'),
        ];
    }

    /**
     * Returns the domain count, or null on CLI error.
     */
    protected function countDomains(VirtualminCliService $virtualmin): ?int
    {
        try {
            $domains = Cache::remember(
                'virtualmin.list_domains',
                self::DOMAIN_CACHE_TTL,
                static fn () => $virtualmin->listDomains(),
            );

            return is_array($domains) ? count($domains) : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveSharedMicroweberVersion(): ?string
    {
        $sharedPath = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');

        foreach (['version.txt', 'VERSION', 'src/version.txt'] as $candidate) {
            $path = $sharedPath.'/'.$candidate;
            if (is_readable($path)) {
                $raw = @file_get_contents($path);
                if (is_string($raw)) {
                    $version = trim(strtok($raw, "\n") ?: '');
                    if ($version !== '') {
                        return substr($version, 0, 32);
                    }
                }
            }
        }

        return null;
    }

    protected function unhealthyDescription(int $disabled, int $errored): string
    {
        if ($disabled === 0 && $errored === 0) {
            return 'all installs healthy';
        }

        $parts = [];
        if ($errored > 0) {
            $parts[] = $errored.' errored';
        }
        if ($disabled > 0) {
            $parts[] = $disabled.' disabled';
        }

        return implode(', ', $parts);
    }
}
