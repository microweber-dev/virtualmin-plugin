<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MicroweberInstallationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Integration test for the /api/virtualmin/webhook end-to-end path:
 * POST → VerifyVirtualminWebhook middleware → VirtualminWebhookController
 * → MicroweberInstallationService. The service is mocked so we assert
 * which lifecycle handler fired without needing the shared-server-
 * scripts installer package.
 *
 * Exercises every rejection reason the middleware can return plus the
 * happy path for each routed event (installed, deleted, modified,
 * enabled, disabled, unknown).
 */
class VirtualminWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected const SECRET = 'unit-test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'virtualmin.webhook_path'        => '/api/virtualmin/webhook',
            'virtualmin.webhook_key'         => self::SECRET,
            'virtualmin.webhook_allowed_ips' => ['127.0.0.1', '::1'],
            'virtualmin.webhook_max_skew'    => 300,
        ]);
    }

    /**
     * Build a valid body + headers combo for the given event payload.
     *
     * @param array<string, mixed> $payload
     * @return array{body: string, headers: array<string, string>}
     */
    protected function signedRequest(array $payload, ?int $timestamp = null, ?string $secret = null): array
    {
        $timestamp ??= time();
        $secret    ??= self::SECRET;

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig  = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        return [
            'body'    => $body,
            'headers' => [
                'Content-Type'        => 'application/json',
                'X-Webhook-Timestamp' => (string) $timestamp,
                'X-Webhook-Signature' => 'sha256=' . $sig,
                'X-Webhook-Key'       => $secret,
            ],
        ];
    }

    protected function mockService(): MockInterface
    {
        return $this->mock(MicroweberInstallationService::class);
    }

    protected function postWebhook(array $headers, string $body): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            method:  'POST',
            uri:     '/api/virtualmin/webhook',
            server:  $this->transformHeadersToServerVars($headers),
            content: $body,
        );
    }

    // --------------------------------------------------------------
    // Middleware rejection paths
    // --------------------------------------------------------------

    public function test_rejects_when_webhook_key_is_not_configured(): void
    {
        config(['virtualmin.webhook_key' => '']);

        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'webhook_key_not_configured');
    }

    public function test_rejects_when_source_ip_is_not_allowed(): void
    {
        config(['virtualmin.webhook_allowed_ips' => ['192.0.2.1']]);

        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'ip_not_allowed');
    }

    public function test_rejects_when_shared_key_header_mismatches(): void
    {
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);
        $signed['headers']['X-Webhook-Key'] = 'wrong-key';

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'webhook_key_mismatch');
    }

    public function test_rejects_when_timestamp_is_missing(): void
    {
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);
        unset($signed['headers']['X-Webhook-Timestamp']);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'timestamp_missing_or_invalid');
    }

    public function test_rejects_when_timestamp_skew_exceeds_max(): void
    {
        // 10 minutes ago, limit is 5 minutes.
        $signed = $this->signedRequest(
            ['event' => 'installed', 'domain' => 'a.test'],
            timestamp: time() - 600,
        );

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'timestamp_skew_exceeded');
    }

    public function test_rejects_when_signature_header_is_missing(): void
    {
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);
        unset($signed['headers']['X-Webhook-Signature']);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'signature_missing');
    }

    public function test_rejects_when_signature_algorithm_is_unsupported(): void
    {
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);
        $signed['headers']['X-Webhook-Signature'] = 'md5=deadbeef';

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'signature_algorithm_unsupported');
    }

    public function test_rejects_when_signature_does_not_match_body(): void
    {
        // Sign with the right key but against a different body — the
        // check should notice because the actual raw body wins.
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);
        $tamperedBody = json_encode(['event' => 'installed', 'domain' => 'evil.test'], JSON_THROW_ON_ERROR);

        $this->postWebhook($signed['headers'], $tamperedBody)
            ->assertStatus(401)
            ->assertJsonPath('reason', 'signature_mismatch');
    }

    // --------------------------------------------------------------
    // Controller validation
    // --------------------------------------------------------------

    public function test_returns_422_when_required_fields_are_missing(): void
    {
        $signed = $this->signedRequest(['event' => '', 'domain' => '']);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    // --------------------------------------------------------------
    // Happy paths — per event routing
    // --------------------------------------------------------------

    public function test_installed_event_routes_to_on_domain_created(): void
    {
        $this->mockService()
            ->shouldReceive('onDomainCreated')
            ->once()
            ->with('a.test', 'alice', '/home/alice', Mockery::any());

        $signed = $this->signedRequest([
            'event'  => 'installed',
            'domain' => 'a.test',
            'user'   => 'alice',
            'home'   => '/home/alice',
        ]);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(200)
            ->assertJson(['status' => 'ok', 'event' => 'installed', 'domain' => 'a.test']);
    }

    public function test_installed_event_forwards_plan_extras_to_service(): void
    {
        $this->mockService()
            ->shouldReceive('onDomainCreated')
            ->once()
            ->with(
                'extras.test',
                'ex',
                '/home/ex',
                Mockery::on(fn ($extras) => is_array($extras)
                    && ($extras['install_type'] ?? null) === 'standalone'
                    && ($extras['db_driver'] ?? null) === 'mysql'
                    && ($extras['language'] ?? null) === 'bg'
                    && ! array_key_exists('event', $extras)
                    && ! array_key_exists('domain', $extras)
                    && ! array_key_exists('timestamp', $extras)),
            );

        $signed = $this->signedRequest([
            'event'        => 'installed',
            'domain'       => 'extras.test',
            'user'         => 'ex',
            'home'         => '/home/ex',
            'install_type' => 'standalone',
            'db_driver'    => 'mysql',
            'language'     => 'bg',
        ]);

        $this->postWebhook($signed['headers'], $signed['body'])->assertStatus(200);
    }

    public function test_deleted_event_routes_to_on_domain_deleted(): void
    {
        $this->mockService()
            ->shouldReceive('onDomainDeleted')
            ->once()
            ->with('bye.test');

        $signed = $this->signedRequest([
            'event'  => 'deleted',
            'domain' => 'bye.test',
        ]);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(200);
    }

    public function test_modified_enabled_disabled_events_all_route_to_on_domain_modified(): void
    {
        $service = $this->mockService();
        $service->shouldReceive('onDomainModified')->times(3);

        foreach (['modified', 'enabled', 'disabled'] as $event) {
            $signed = $this->signedRequest([
                'event'  => $event,
                'domain' => 'm.test',
                'user'   => 'm',
                'home'   => '/home/m',
            ]);

            $this->postWebhook($signed['headers'], $signed['body'])
                ->assertStatus(200)
                ->assertJsonPath('event', $event);
        }
    }

    public function test_unknown_event_acks_200_without_dispatching(): void
    {
        $service = $this->mockService();
        // None of the lifecycle methods should be called.
        $service->shouldNotReceive('onDomainCreated');
        $service->shouldNotReceive('onDomainDeleted');
        $service->shouldNotReceive('onDomainModified');

        $signed = $this->signedRequest([
            'event'  => 'totally-new-event-type',
            'domain' => 'future.test',
        ]);

        $this->postWebhook($signed['headers'], $signed['body'])
            ->assertStatus(200)
            ->assertJsonPath('event', 'totally-new-event-type');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
