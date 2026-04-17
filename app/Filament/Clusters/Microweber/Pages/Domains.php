<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Models\MicroweberInstallation;
use App\Services\VirtualminCliService;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Virtualmin Domains — Filament landing page.
 *
 * Lists every domain the `virtualmin list-domains` CLI returns and
 * cross-references it with `microweber_installations` so an operator
 * can see, at a glance, which virtual servers have the Microweber
 * feature deployed and which are still waiting (or have errored).
 *
 * The heavy lifting lives in VirtualminCliService::listDomains and
 * MicroweberInstallation scopes. This page just fans the two data
 * sources into a single array of rows the view renders as a table.
 */
class Domains extends Page
{
    /**
     * Possible per-domain status values surfaced in the table.
     *
     * - installed : active MicroweberInstallation record for the domain
     * - disabled  : installation exists but is suspended
     * - error     : last install attempt failed; record retained for retry
     * - none      : domain exists in Virtualmin but has no MW record yet
     */
    public const STATUS_INSTALLED = 'installed';
    public const STATUS_DISABLED  = 'disabled';
    public const STATUS_ERROR     = 'error';
    public const STATUS_NONE      = 'none';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Virtualmin Domains';

    protected static ?string $title = 'Virtualmin Domains';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.clusters.microweber.pages.domains';

    /**
     * Rows handed to the blade view. Populated once on mount so the
     * view doesn't re-shell out per render.
     *
     * @var array<int, array{domain: string, status: string, installation: ?MicroweberInstallation}>
     */
    public array $rows = [];

    public function mount(VirtualminCliService $virtualmin): void
    {
        $domains = $virtualmin->listDomains();

        // Eager-load the matching MW installation records keyed by domain
        // so we touch the DB exactly once instead of per row.
        $installations = MicroweberInstallation::query()
            ->whereIn('domain_name', $domains)
            ->get()
            ->keyBy('domain_name');

        $rows = [];
        foreach ($domains as $domain) {
            $installation = $installations->get($domain);
            $rows[] = [
                'domain'       => $domain,
                'status'       => $this->resolveStatus($installation),
                'installation' => $installation,
            ];
        }

        $this->rows = $rows;
    }

    protected function resolveStatus(?MicroweberInstallation $installation): string
    {
        if ($installation === null) {
            return self::STATUS_NONE;
        }

        return match ($installation->status) {
            MicroweberInstallation::STATUS_ACTIVE   => self::STATUS_INSTALLED,
            MicroweberInstallation::STATUS_DISABLED => self::STATUS_DISABLED,
            MicroweberInstallation::STATUS_ERROR    => self::STATUS_ERROR,
            default                                 => self::STATUS_NONE,
        };
    }
}
