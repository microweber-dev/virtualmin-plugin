<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\QueueJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Pins the Queue Filament resource: route registration, model wiring,
 * and the JSON-payload→displayName accessor used by the table column.
 *
 * The resource is the operator's "is the queue draining?" view; if a
 * future refactor removes it, every domain-create that quietly fails
 * to fire its webhook becomes invisible until someone SSHes.
 */
class QueueJobResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_route_is_registered(): void
    {
        $this->assertTrue(Route::has('filament.admin.resources.queue-jobs.index'));
    }

    public function test_authed_user_can_load_the_index_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)
            ->get(route('filament.admin.resources.queue-jobs.index'))
            ->assertOk();
    }

    public function test_display_name_accessor_pulls_from_payload_json(): void
    {
        DB::table('jobs')->insert([
            'queue'        => 'default',
            'payload'      => json_encode(['displayName' => 'App\Jobs\DownloadMicroweber']),
            'attempts'     => 0,
            'reserved_at'  => null,
            'available_at' => time(),
            'created_at'   => time(),
        ]);

        $job = QueueJob::first();

        $this->assertSame('App\Jobs\DownloadMicroweber', $job->display_name);
        $this->assertSame('pending', $job->status);
    }

    public function test_status_accessor_reflects_reserved_and_delayed_state(): void
    {
        DB::table('jobs')->insert([
            'queue'        => 'default',
            'payload'      => json_encode(['displayName' => 'X']),
            'attempts'     => 1,
            'reserved_at'  => time(),
            'available_at' => time(),
            'created_at'   => time(),
        ]);
        DB::table('jobs')->insert([
            'queue'        => 'default',
            'payload'      => json_encode(['displayName' => 'Y']),
            'attempts'     => 0,
            'reserved_at'  => null,
            'available_at' => time() + 600,
            'created_at'   => time(),
        ]);

        $jobs = QueueJob::orderBy('id')->get();
        $this->assertSame('in_flight', $jobs[0]->status);
        $this->assertSame('delayed',   $jobs[1]->status);
    }
}
