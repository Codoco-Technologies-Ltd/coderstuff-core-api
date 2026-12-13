<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_answers_without_any_dependency(): void
    {
        DB::shouldReceive('select')->never();
        Redis::shouldReceive('connection')->never();

        $this->get('/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_ready_when_database_and_redis_answer(): void
    {
        DB::shouldReceive('select')->once()->andReturn([]);
        Redis::shouldReceive('connection->command')->once()->andReturn(true);

        $this->get('/ready')->assertOk()->assertExactJson([
            'status' => 'ok',
            'checks' => ['database' => 'ok', 'redis' => 'ok'],
        ]);
    }

    public function test_not_ready_names_the_failed_dependency_without_leaking_the_error(): void
    {
        DB::shouldReceive('select')->once()->andThrow(new RuntimeException('secret-detail'));
        Redis::shouldReceive('connection->command')->once()->andReturn(true);

        $this->get('/ready')
            ->assertStatus(503)
            ->assertJsonPath('checks.database', 'fail')
            ->assertJsonPath('checks.redis', 'ok')
            ->assertDontSee('secret-detail');
    }

    public function test_unknown_routes_answer_in_json(): void
    {
        $this->get('/nope')->assertNotFound()->assertJsonStructure(['message']);
    }
}
