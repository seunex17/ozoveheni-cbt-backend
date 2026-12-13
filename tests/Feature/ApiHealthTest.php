<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['cache.stores.file' => ['driver' => 'array']]);
});

test('public API health verifies the database once and returns its exact identity without credentials or an accept header', function () {
    DB::shouldReceive('select')->once()->with('SELECT 1')->andReturn([(object) ['1' => 1]]);
    $this->get('/api/health')->assertOk()->assertExactJson([
        'service' => 'ozoveheni-exam-api', 'status' => 'ok',
    ])->assertHeader('Content-Type', 'application/json')->assertHeader('Cache-Control', 'no-store, private');
});

test('API health reports database failure as 503 without exposing connection details', function () {
    $error = new RuntimeException('Database password secret-value connection failure');
    DB::shouldReceive('select')->once()->with('SELECT 1')->andThrow($error);
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with($error);
    $this->get('/api/health')->assertServiceUnavailable()->assertExactJson([
        'service' => 'ozoveheni-exam-api', 'status' => 'unavailable',
    ])->assertHeader('Cache-Control', 'no-store, private');
});

test('health checks are rate limited without querying the database after the limit', function () {
    DB::shouldReceive('select')->times(60)->with('SELECT 1')->andReturn([(object) ['1' => 1]]);
    for ($request = 0; $request < 60; $request++) {
        $this->getJson('/api/health')->assertOk();
    }
    $this->getJson('/api/health')->assertTooManyRequests()->assertHeader('Retry-After');
});
