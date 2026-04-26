<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MicroweberInstallation;
use Illuminate\Console\Command;

/**
 * Read-only CLI display of `microweber_installations`.
 *
 * Distinct from `microweber:scan-installations` (which walks the
 * filesystem and reconciles DB state — a write operation). This
 * command just prints what the dashboard already knows, in a
 * tabular form ops can grep / pipe to awk / paste into tickets.
 *
 * Output formats:
 *   table  — the default, human-readable
 *   json   — array of objects, one per row, for scripted callers
 *   csv    — minimal CSV for spreadsheets
 */
class ListInstallations extends Command
{
    protected $signature = 'microweber:list-installations
                            {--status=        : Filter by status (active, disabled, error)}
                            {--domain=        : Filter by domain (substring match)}
                            {--format=table   : Output format (table | json | csv)}';

    protected $description = 'Print the microweber_installations table';

    public function handle(): int
    {
        $query = MicroweberInstallation::query();

        if ($status = (string) $this->option('status')) {
            $query->where('status', $status);
        }
        if ($domain = (string) $this->option('domain')) {
            $query->where('domain_name', 'like', '%' . $domain . '%');
        }

        $rows = $query->orderBy('id')->get([
            'id', 'domain_name', 'system_username', 'status',
            'installation_type', 'installation_path', 'created_at',
        ])->map(fn ($r) => [
            'id'                => $r->id,
            'domain_name'       => $r->domain_name,
            'system_username'   => $r->system_username,
            'status'            => $r->status,
            'installation_type' => $r->installation_type,
            'installation_path' => $r->installation_path,
            'created_at'        => optional($r->created_at)->format('Y-m-d H:i'),
        ])->all();

        if ($rows === []) {
            $this->info('No installations found.');
            return self::SUCCESS;
        }

        $format = strtolower((string) $this->option('format'));
        match ($format) {
            'json'  => $this->line(json_encode($rows, JSON_PRETTY_PRINT)),
            'csv'   => $this->emitCsv($rows),
            default => $this->table(array_keys($rows[0]), $rows),
        };

        return self::SUCCESS;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    protected function emitCsv(array $rows): void
    {
        $headers = array_keys($rows[0]);
        $this->line(implode(',', $headers));
        foreach ($rows as $row) {
            $this->line(implode(',', array_map(
                static fn ($v) => '"' . str_replace('"', '""', (string) $v) . '"',
                $row,
            )));
        }
    }
}
