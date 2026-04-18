<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Services\VirtualminCliService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only view over live Virtualmin domains.
 *
 *   GET /api/domains              → list via `virtualmin list-domains`
 *   GET /api/domains/{domain}     → detail via `virtualmin info-domain`
 *
 * Replaces PhyrePanel's CRUD over its own `domains` table with a
 * reflection of what Virtualmin actually has. Write operations
 * (create/delete) are intentionally not exposed — Virtualmin IS the
 * source of truth for domain state; operators use Webmin or
 * `virtualmin create-domain` to mutate.
 */
class DomainsController extends ApiController
{
    public function __construct(protected VirtualminCliService $virtualmin) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $domains = $this->virtualmin->listDomains();
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: ' . $e->getMessage(), 502);
        }

        if ($filter = trim((string) $request->query('domain', ''))) {
            $domains = array_values(array_filter(
                $domains,
                static fn (string $d): bool => $d === $filter,
            ));
        }

        return $this->ok('Domains found', [
            'domains' => $domains,
            'count'   => count($domains),
        ]);
    }

    public function show(string $domain): JsonResponse
    {
        try {
            $info = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: ' . $e->getMessage(), 502);
        }

        if (!$info) {
            return $this->error('Domain not found', 404);
        }

        return $this->ok('Domain found', ['domain' => $info]);
    }
}
