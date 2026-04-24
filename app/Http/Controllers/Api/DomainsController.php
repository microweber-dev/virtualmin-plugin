<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Jobs\CreateVirtualminDomainJob;
use App\Services\VirtualminCliService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Live view + write over Virtualmin domains.
 *
 *   GET    /api/domains              → list via `virtualmin list-domains`
 *   GET    /api/domains/{domain}     → detail via `virtualmin info-domain`
 *   POST   /api/domains              → create via `virtualmin create-domain`
 *   DELETE /api/domains/{domain}     → delete via `virtualmin delete-domain`
 *
 * Mirrors PhyrePanel's hosting-subscription CRUD shape so existing
 * integrations can drive site provisioning over HTTP. Virtualmin is
 * still the source of truth — every write call is a `virtualmin`
 * shell-out, not a synthesized DB row. The Microweber feature is
 * enabled by default on create (`with_microweber=true`); the
 * plugin's `feature_setup` then runs `install-microweber.sh`,
 * switches the domain to fcgid, and notifies the dashboard.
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

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'domain'           => ['required', 'string', 'regex:/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/i', 'max:253'],
            'password'         => ['required', 'string', 'min:8', 'max:255'],
            'plan'             => ['nullable', 'string', 'max:128'],
            'description'      => ['nullable', 'string', 'max:255'],
            'with_microweber'  => ['nullable', 'boolean'],
            'mail'             => ['nullable', 'boolean'],
            'mysql'            => ['nullable', 'boolean'],
            'dns'              => ['nullable', 'boolean'],
            'web'              => ['nullable', 'boolean'],
            'unix'             => ['nullable', 'boolean'],
            'dir'              => ['nullable', 'boolean'],
            'default_features' => ['nullable', 'boolean'],
        ]);

        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $extra = [
            'mail'             => $request->boolean('mail', true),
            'mysql'            => $request->boolean('mysql', true),
            'dns'              => $request->boolean('dns', true),
            'web'              => $request->boolean('web', true),
            'unix'             => $request->boolean('unix', true),
            'dir'              => $request->boolean('dir', true),
            'default-features' => $request->boolean('default_features', true),
        ];

        if ($request->boolean('with_microweber', true)) {
            $extra['virtualmin-microweber'] = true;
        }
        if ($plan = $request->input('plan')) {
            $extra['plan'] = $plan;
        }
        if ($desc = $request->input('description')) {
            $extra['desc'] = $desc;
        }

        // Dispatch via the queue worker (php-cli) instead of running
        // sync. `virtualmin create-domain` triggers a system-wide
        // php-fpm restart mid-flight to register the new pool, which
        // would kill our HTTP request → 502. The supervisor-managed
        // queue worker is on php-cli and survives that restart.
        $domain = $request->string('domain')->toString();
        CreateVirtualminDomainJob::dispatch($domain, $request->string('password')->toString(), $extra);

        return $this->ok(
            'Domain create queued',
            [
                'domain'         => $domain,
                'status'         => 'accepted',
                'check_progress' => route('api.installations.index', ['domain' => $domain]),
                'note'           => 'Poll the check_progress URL; the dashboard records a microweber_installations row once the plugin webhook fires (typically 30-60s after dispatch).',
            ],
            202,
        );
    }

    public function destroy(string $domain): JsonResponse
    {
        try {
            $existing = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: ' . $e->getMessage(), 502);
        }

        if (!$existing) {
            return $this->error('Domain not found', 404);
        }

        try {
            $result = $this->virtualmin->deleteDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: ' . $e->getMessage(), 502);
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            return $this->error(
                'Domain delete failed: ' . (string) ($result['error'] ?? $result['output'] ?? 'unknown'),
                502,
                ['result' => $result],
            );
        }

        return $this->ok('Domain deleted', ['domain' => $domain]);
    }
}
