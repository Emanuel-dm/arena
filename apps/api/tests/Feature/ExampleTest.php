<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_returns_service_json(): void
    {
        $this->get('/')
            ->assertStatus(200)
            ->assertJson(['service' => 'arena-api', 'phase' => '00']);
    }

    public function test_health_endpoint_up(): void
    {
        $this->get('/up')->assertStatus(200);
    }
}
