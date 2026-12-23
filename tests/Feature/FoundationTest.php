<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    public function test_health_reports_migrated_database_and_request_id(): void
    {
        $response = $this->getJson('/api/v1/health', ['X-Request-ID' => 'not-trusted']);
        $response->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertNotEmpty($response->headers->get('X-Request-ID'));
        $this->assertNotSame('not-trusted', $response->headers->get('X-Request-ID'));
    }

    public function test_health_is_unavailable_without_foundation_tables(): void
    {
        Schema::shouldReceive('hasTable')->with('migrations')->once()->andReturn(false);
        $response = $this->getJson('/api/v1/health');
        $response->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        $this->assertSame($response->headers->get('X-Request-ID'), $response->json('request_id'));
    }

    public function test_health_rejects_an_unapplied_release_migration(): void
    {
        DB::beginTransaction();
        try {
            DB::table('migrations')->where('migration', '2026_12_23_000006_add_document_language')->delete();
            $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        } finally {
            DB::rollBack();
        }
        $this->getJson('/api/v1/health')->assertOk();
    }

    public function test_missing_api_route_has_a_correlated_json_error(): void
    {
        $response = $this->get('/api/v1/not-implemented-yet');
        $response->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->assertSame($response->headers->get('X-Request-ID'), $response->json('request_id'));
    }

    public function test_sanctum_csrf_endpoint_is_mounted(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
    }
}
