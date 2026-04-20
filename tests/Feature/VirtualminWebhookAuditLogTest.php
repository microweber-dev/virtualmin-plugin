<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\VirtualminWebhookLog;
use App\Services\MicroweberInstallationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Pins the audit-log writes added in Phase 14.
 *
 * The migration creates `virtualmin_webhook_logs` and PLAN/04
 * promises an audit trail; before this fix nothing wrote to the
 * table. These tests assert that:
 *
 *   - middleware rejections persist a row with status=rejected
 *     and the `reason=` code in `error`
 *   - controller's missing-required-fields branch persists status=
 *     rejected with `error=missing_required_fields`
 *   - happy-path requests transition received → processed in a
 *     SINGLE row (not two)
 *   - service-handler exceptions transition received → failed and
 *     copy the exception message into `error`
 */
class VirtualminWebhookAuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected const SECRET = 'audit-log-test-secret';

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

    /** @param array<string, mixed> $payload */
    protected function signedRequest(array $payload): array
    {
        $timestamp = time();
        $body      = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig       = hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);

        return [
            'body'    => $body,
            'headers' => [
                'Content-Type'        => 'application/json',
                'X-Webhook-Timestamp' => (string) $timestamp,
                'X-Webhook-Signature' => 'sha256=' . $sig,
                'X-Webhook-Key'       => self::SECRET,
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

    public function test_middleware_rejection_writes_a_rejected_row(): void
    {
        config(['virtualmin.webhook_allowed_ips' => ['10.0.0.1']]);   // not us
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);

        $this->postWebhook($signed['headers'], $signed['body'])->assertStatus(401);

        $this->assertSame(1, VirtualminWebhookLog::query()->count());
        $row = VirtualminWebhookLog::first();
        $this->assertSame(VirtualminWebhookLog::STATUS_REJECTED, $row->status);
        $this->assertSame('ip_not_allowed', $row->error);
        $this->assertSame('installed', $row->event);
        $this->assertSame('a.test', $row->domain);
        $this->assertIsArray($row->payload);
        $this->assertSame('a.test', $row->payload['domain'] ?? null);
    }

    public function test_signature_mismatch_writes_a_rejected_row_with_the_reason(): void
    {
        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);
        // Mutate the body after signing so the HMAC no longer matches.
        $tampered = str_replace('a.test', 'a.evil.test', $signed['body']);

        $this->postWebhook($signed['headers'], $tampered)->assertStatus(401);

        $row = VirtualminWebhookLog::first();
        $this->assertSame(VirtualminWebhookLog::STATUS_REJECTED, $row->status);
        $this->assertSame('signature_mismatch',                 $row->error);
    }

    public function test_missing_required_fields_writes_a_rejected_row(): void
    {
        // Valid signature, valid timestamp, valid IP — but no `event`.
        $signed = $this->signedRequest(['domain' => 'a.test']);

        $this->postWebhook($signed['headers'], $signed['body'])->assertStatus(422);

        $row = VirtualminWebhookLog::first();
        $this->assertSame(VirtualminWebhookLog::STATUS_REJECTED,  $row->status);
        $this->assertSame('missing_required_fields',              $row->error);
    }

    public function test_happy_path_transitions_received_to_processed_in_one_row(): void
    {
        $this->mockService()->shouldReceive('onDomainCreated')->once()
            ->with('a.test', 'auser', '/home/auser', Mockery::any());

        $signed = $this->signedRequest([
            'event'  => 'installed',
            'domain' => 'a.test',
            'user'   => 'auser',
            'home'   => '/home/auser',
        ]);

        $this->postWebhook($signed['headers'], $signed['body'])->assertOk();

        $this->assertSame(1, VirtualminWebhookLog::query()->count(),
            'controller must update the existing row, not insert a second');
        $row = VirtualminWebhookLog::first();
        $this->assertSame(VirtualminWebhookLog::STATUS_PROCESSED, $row->status);
        $this->assertNull($row->error);
        $this->assertSame('auser',         $row->user);
        $this->assertSame('/home/auser',   $row->home);
    }

    public function test_handler_exception_transitions_received_to_failed_with_message(): void
    {
        $this->mockService()->shouldReceive('onDomainCreated')->once()
            ->andThrow(new RuntimeException('installer blew up'));

        $signed = $this->signedRequest(['event' => 'installed', 'domain' => 'a.test']);

        // The endpoint still returns 200 — the plugin would otherwise
        // retry against a permanent fault. The audit row carries the
        // failure for the operator to see.
        $this->postWebhook($signed['headers'], $signed['body'])->assertOk();

        $row = VirtualminWebhookLog::first();
        $this->assertSame(VirtualminWebhookLog::STATUS_FAILED, $row->status);
        $this->assertStringContainsString('installer blew up', (string) $row->error);
    }
}
