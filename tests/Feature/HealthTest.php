<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
class HealthTest extends TestCase
{
    use RefreshDatabase;
    public function test_health_endpoint_returns_ok(): void
    {
        $this->getJson('/api/health')->assertOk()->assertExactJson(['status'=>'ok']);
        $this->getJson('/health')->assertOk()->assertExactJson(['status'=>'ok']);
    }
}
